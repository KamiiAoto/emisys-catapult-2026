<script setup>
// 右下の丸い「？」。押すと、絵の使い方と、困ったときの答えが出る
import { nextTick, ref } from 'vue';
import { arrowKey } from '../../utils/shortcutKey';
import AnswerDialog from './AnswerDialog.vue';

const FAQ = [
    ['当てはまる選択肢がない', '「その他・補足」に入力してください。選択肢を選ばなくても送信できます。'],
    ['回答を修正したい', '送信前であれば、付箋を開いて修正できます。「送信」の中にある付箋は、押すと元の場所に戻ります。'],
    ['すぐに回答できない質問がある', '回答できた分だけ、先に送信できます。残りは、期限までに同じリンクから回答してください。'],
    ['途中でページを閉じてしまった', '同じ端末とブラウザで、もう一度リンクを開いてください。お名前以外の入力内容は残っています。'],
    ['送信できない', '通信環境を確認して、もう一度送信してください。入力した回答は残っています。'],
    ['期限を過ぎた・送信後に修正したい', '開発担当者にお問い合わせください。'],
];

// キーの一覧は、マウスのある端末（キーボードのある PC）だけに出す。Windows は Ctrl、Mac は ⌘（Mac の Ctrl も効く）
const KEYS = [
    [['←', '↓', '↑', '→'], '移動'],
    [['h', 'j', 'k', 'l'], '移動'],
    [['Enter'], '開く'],
    [['Shift', '+', '矢印'], '付箋を動かす'],
    [['Shift', '+', 'Enter'], '重なった付箋をまとめる'],
    [['1', '〜', '9'], '選択肢を選ぶ'],
    [['Ctrl', '/', '⌘', '+', 'Enter'], '送信内容を開く・送信'],
    [['Esc'], '閉じる'],
    [['?'], '使い方を開く'],
];

const isTouch = window.matchMedia('(pointer: coarse)').matches;

const open = ref(false);
defineExpose({
    show: () => {
        open.value = true;
    },
});
const buttonEl = ref(null);

// 困ったときの答えを、上下のキー（k・j も同じ）で移る。Enter で開くのは summary のもとの動き。いちばん上は見出しに戻る
function onKeydown(event) {
    const arrow = arrowKey(event);
    if (!['ArrowUp', 'ArrowDown'].includes(arrow)) {
        return;
    }
    event.preventDefault();
    const stops = [...event.currentTarget.querySelectorAll('h2, summary')];
    const index = Math.max(0, stops.indexOf(event.target));
    stops[index + (arrow === 'ArrowDown' ? 1 : -1)]?.focus();
}

async function close() {
    open.value = false;
    await nextTick();
    buttonEl.value.focus({ preventScroll: true });
}
</script>

<template>
    <button
        ref="buttonEl"
        type="button"
        class="ask"
        aria-label="使い方"
        aria-haspopup="dialog"
        @click="open = true"
    >
        ?
    </button>
    <AnswerDialog
        v-if="open"
        class="help"
        title="使い方"
        @keydown="onKeydown"
        @close="close"
    >
        <ol class="steps">
            <li>
                <svg
                    viewBox="0 0 100 84"
                    aria-hidden="true"
                >
                    <path
                        d="M14 10h72v64h-72z"
                        fill="var(--note)"
                    />
                    <path
                        d="M14 10h72v7h-72z"
                        fill="#00000018"
                    />
                    <path
                        d="M22 24h44M22 30h28"
                        stroke="var(--ink)"
                        stroke-width="2.5"
                    />
                    <path
                        d="M22 38h56v9h-56z"
                        fill="var(--answer)"
                    />
                    <path
                        d="M22 50h56v9h-56z"
                        fill="var(--answer)"
                    />
                    <path
                        d="M22 50h56v9h-56z"
                        fill="none"
                        stroke="var(--ink)"
                        stroke-width="2"
                    />
                    <path
                        d="M22 62h56v8h-56z"
                        fill="var(--answer)"
                    />
                    <g class="finger">
                        <path
                            d="M62 53c0-5 7-5 7 0v11l9 2c4 1 5 3 4 7l-2 9h-15l-9-12c-2-3 1-6 4-4l2 2z"
                            fill="#fff"
                            stroke="var(--ink)"
                            stroke-width="1.8"
                            stroke-linejoin="round"
                        />
                    </g>
                </svg>
                付箋に回答
            </li>
            <li>
                <svg
                    viewBox="0 0 100 84"
                    aria-hidden="true"
                >
                    <path
                        d="M8 40h30v30h-30z"
                        fill="var(--note)"
                    />
                    <path
                        d="M8 40h30v5h-30z"
                        fill="#00000018"
                    />
                    <path
                        d="M13 58h22v9h-22z"
                        fill="var(--answer)"
                    />
                    <path
                        d="M44 46h30v30h-30z"
                        fill="var(--note)"
                    />
                    <path
                        d="M44 46h30v5h-30z"
                        fill="#00000018"
                    />
                    <path
                        d="M49 64h22v9h-22z"
                        fill="var(--answer)"
                    />
                    <path
                        d="M52 15v-5h16v5h24v26h-40z"
                        fill="var(--folder)"
                    />
                    <g class="finger">
                        <path
                            d="M68 24c0-5 7-5 7 0v11l9 2c4 1 5 3 4 7l-2 9h-15l-9-12c-2-3 1-6 4-4l2 2z"
                            fill="#fff"
                            stroke="var(--ink)"
                            stroke-width="1.8"
                            stroke-linejoin="round"
                        />
                    </g>
                </svg>
                「送信」を押す
            </li>
            <li>
                <svg
                    viewBox="0 0 100 84"
                    aria-hidden="true"
                >
                    <path
                        d="M12 8h76v68h-76z"
                        fill="var(--folder)"
                    />
                    <path
                        d="M20 15h60v13h-60z"
                        fill="var(--note)"
                    />
                    <path
                        d="M44 18h32v7h-32z"
                        fill="var(--answer)"
                    />
                    <path
                        d="M20 33h60v13h-60z"
                        fill="var(--note)"
                    />
                    <path
                        d="M44 36h32v7h-32z"
                        fill="var(--answer)"
                    />
                    <path
                        d="M20 54h60v15h-60z"
                        fill="var(--note)"
                    />
                    <path
                        d="M41 61.5h15M51 57l5 4.5-5 4.5"
                        fill="none"
                        stroke="var(--ink)"
                        stroke-width="2.5"
                    />
                    <g class="finger">
                        <path
                            d="M62 52c0-5 7-5 7 0v11l9 2c4 1 5 3 4 7l-2 9h-15l-9-12c-2-3 1-6 4-4l2 2z"
                            fill="#fff"
                            stroke="var(--ink)"
                            stroke-width="1.8"
                            stroke-linejoin="round"
                        />
                    </g>
                </svg>
                確認して送信
            </li>
        </ol>
        <ol class="steps more">
            <li>
                <svg
                    viewBox="0 0 100 84"
                    aria-hidden="true"
                >
                    <path
                        d="M10 40h32v32h-32z"
                        fill="none"
                        stroke="var(--ink)"
                        stroke-dasharray="4 3"
                        stroke-width="1.5"
                    />
                    <g
                        class="carry"
                        style="--from: -46px 26px"
                    >
                        <path
                            d="M56 14h32v32h-32z"
                            fill="var(--note)"
                        />
                        <path
                            d="M56 14h32v5h-32z"
                            fill="#00000018"
                        />
                        <path
                            d="M70 30c0-5 7-5 7 0v11l9 2c4 1 5 3 4 7l-2 9h-15l-9-12c-2-3 1-6 4-4l2 2z"
                            fill="#fff"
                            stroke="var(--ink)"
                            stroke-width="1.8"
                            stroke-linejoin="round"
                        />
                    </g>
                </svg>
                {{ isTouch ? '長押しして動かす' : 'つかんで動かす' }}
            </li>
            <li>
                <svg
                    viewBox="0 0 100 84"
                    aria-hidden="true"
                >
                    <path
                        d="M33 14h36v10h-36z"
                        fill="#fff"
                    />
                    <path
                        d="M33 24h36v34h-36z"
                        fill="var(--note)"
                    />
                    <g
                        class="carry"
                        style="--from: 20px 14px"
                    >
                        <path
                            d="M33 38h36v34h-36z"
                            fill="var(--note)"
                        />
                        <path
                            d="M33 38h36v5h-36z"
                            fill="#00000018"
                        />
                        <path
                            d="M52 48c0-5 7-5 7 0v11l9 2c4 1 5 3 4 7l-2 9h-15l-9-12c-2-3 1-6 4-4l2 2z"
                            fill="#fff"
                            stroke="var(--ink)"
                            stroke-width="1.8"
                            stroke-linejoin="round"
                        />
                    </g>
                </svg>
                重ねてまとめる
            </li>
        </ol>
        <dl class="keys">
            <div
                v-for="[keys, action] in KEYS"
                :key="keys.join()"
            >
                <dt>
                    <component
                        :is="['〜', '/', '+'].includes(key) ? 'span' : 'kbd'"
                        v-for="key in keys"
                        :key="key"
                    >
                        {{ key }}
                    </component>
                </dt>
                <dd>{{ action }}</dd>
            </div>
        </dl>
        <details
            v-for="[question, answer] in FAQ"
            :key="question"
            name="answer-faq"
        >
            <summary>{{ question }}</summary>
            <p>{{ answer }}</p>
        </details>
    </AnswerDialog>
</template>

<style scoped>
.ask {
    position: fixed;
    right: 16px;
    bottom: 16px;
    z-index: 18;
    width: 48px;
    height: 48px;
    border-radius: 50%;
    background: #fff;
    font-size: 1.5rem;
    font-weight: 700;
    line-height: 1;
    box-shadow: 0 0 0 2px var(--ink), 0 8px 12px -4px rgb(30 30 28 / 0.6);
}

.help {
    background: #fff;
}

.steps {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 10px;
    margin-block: 16px 22px;
}

.steps li {
    position: relative;
    font-size: 0.8125rem;
    font-weight: 700;
    line-height: 1.4;
    text-align: center;
}

.steps svg {
    display: block;
    width: 100%;
    margin-bottom: 6px;
    background: var(--wall);
}

.more {
    grid-template-columns: repeat(2, minmax(0, 1fr));
    margin-top: 0;
}

.more svg {
    width: 66%;
    margin-inline: auto;
}

.steps:not(.more) li + li::before {
    content: '';
    position: absolute;
    top: 32%;
    left: -9px;
    border: 6px solid transparent;
    border-right: 0;
    border-left: 8px solid var(--ink);
}

@media (prefers-reduced-motion: no-preference) {
    .finger {
        animation: press 1.6s 2 both;
    }

    .carry {
        animation: carry 1.6s 2 both;
    }
}

@keyframes press {
    0% { translate: 14px 16px; }
    45%, 60%, 100% { translate: 0 0; }
    70% { translate: 0 3px; }
}

@keyframes carry {
    0%, 20% { translate: var(--from); }
    80%, 100% { translate: 0 0; }
}

.keys {
    display: none;
    grid-template-columns: repeat(auto-fit, minmax(min(100%, 9rem), 1fr));
    gap: 8px 16px;
    margin-bottom: 22px;
    font-size: 0.875rem;
}

@media (hover: hover) and (pointer: fine) {
    .keys {
        display: grid;
    }
}

.keys div {
    display: flex;
    flex-wrap: wrap;
    gap: 4px 10px;
    align-items: center;
}

.keys dt {
    display: flex;
    flex-wrap: wrap;
    gap: 3px;
}

kbd {
    min-width: 1.75rem;
    padding: 1px 6px;
    border: 1px solid var(--ink);
    border-bottom-width: 3px;
    font: inherit;
    font-weight: 700;
    text-align: center;
}

details {
    border-top: 1px solid rgb(30 30 28 / 0.33);
}

details:last-of-type {
    border-bottom: 1px solid rgb(30 30 28 / 0.33);
}

summary {
    position: relative;
    min-height: 48px;
    padding: 10px 32px 10px 2px;
    font-weight: 700;
    cursor: pointer;
    list-style: none;
}

summary::-webkit-details-marker {
    display: none;
}

summary::after {
    content: '';
    position: absolute;
    top: 18px;
    right: 10px;
    width: 9px;
    height: 9px;
    border: solid var(--ink);
    border-width: 0 2.5px 2.5px 0;
    rotate: 45deg;
}

[open] > summary::after {
    top: 23px;
    rotate: 225deg;
}

details p {
    margin-bottom: 14px;
    padding: 8px 14px;
    background: var(--answer);
}
</style>

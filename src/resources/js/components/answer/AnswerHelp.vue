<script setup>
// 右下の丸い「？」。押すと、絵の使い方と、困ったときの答えが出る
import { nextTick, ref } from 'vue';
import AnswerDialog from './AnswerDialog.vue';

const FAQ = [
    ['合う選択肢がない', '「ひとこと」に書いてください。'],
    ['答えを直したい', '付箋をもう一度押して、選び直してください。フォルダの中の付箋は、押すと壁に戻ります。'],
    ['すぐに答えられない質問がある', '答えた分だけ、先に送れます。残りは、同じリンクから後で送ってください。'],
    ['途中で閉じてしまった', '同じ端末で、同じリンクを開いてください。答えは残っています。'],
    ['「送れませんでした」と出た', '電波を確かめて、もう一度「送る」を押してください。'],
    ['期限が過ぎた・送った答えを変えたい', '開発者にご連絡ください。'],
];

const open = ref(false);
const buttonEl = ref(null);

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
                押して選ぶ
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
                フォルダを押す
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
                送る
            </li>
        </ol>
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
    box-shadow: 0 0 0 2px var(--ink), 0 8px 12px -4px #14211f99;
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

.steps li + li::before {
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
}

@keyframes press {
    0% { translate: 14px 16px; }
    45%, 60%, 100% { translate: 0 0; }
    70% { translate: 0 3px; }
}

details {
    border-top: 1px solid #14211f55;
}

details:last-of-type {
    border-bottom: 1px solid #14211f55;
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

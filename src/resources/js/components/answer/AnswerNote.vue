<script setup>
// 貼ってある付箋 1 枚（ボードにそのまま置いた物と、束の中の物）。大きさは --w・--h・--strip（AnswerBoard）で決まる
import { answerText, hasAnswer, isDead } from '../../composables/useAnswerBoard';

defineProps({
    note: { type: Object, required: true },
    number: { type: Number, required: true },
    until: { type: String, default: '' },
    // 束の中で、ほかの付箋の下になっている。上の端だけが見える
    covered: { type: Boolean, default: false },
});
defineEmits(['open']);

const TAGS = { expired: '期限切れ', answered: '回答済み', arrived: '回答済み', closed: '取り下げ', link: '送信不可' };
</script>

<template>
    <li
        class="note"
        :class="{ dead: isDead(note), covered, answered: hasAnswer(note), dated: until }"
        :style="{ viewTransitionName: `note-${note.id}` }"
        :data-grab="`note:${note.id}`"
    >
        <button
            type="button"
            :data-note="note.id"
            aria-haspopup="dialog"
            @click="$emit('open', note, $event)"
        >
            <span
                v-if="isDead(note)"
                class="tag"
            >{{ TAGS[note.err] }}</span>
            <span class="question">{{ number }}．{{ note.question }}</span>
            <span
                v-if="until && !isDead(note)"
                class="until"
            >{{ until }} まで</span>
            <span
                v-if="hasAnswer(note)"
                class="answer"
                :data-answer="covered ? undefined : ''"
            ><span>{{ answerText(note) }}</span></span>
        </button>
    </li>
</template>

<style scoped>
.note {
    position: relative;
    display: flex;
    width: var(--w);
    height: var(--h);
    background: var(--note);
    box-shadow: 0 1px 0 #0002, 0 14px 14px -10px rgb(30 30 28 / 0.5);
}

.note:hover {
    box-shadow: 0 1px 0 #0002, 0 20px 18px -10px rgb(30 30 28 / 0.6);
}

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

button {
    /* キーで移ったとき、右上のフォルダの下に隠れない位置まで動かす */
    scroll-margin: 110px 0 24px;
    display: flex;
    flex: 1;
    flex-direction: column;
    gap: 6px;
    min-width: 0;
    padding: 36px 14px 12px;
    overflow: hidden;
    font-weight: 700;
    line-height: 1.5;
    text-align: start;
    overflow-wrap: anywhere;
}

button:focus-visible {
    outline-offset: -4px;
}

.question,
.answer span {
    display: -webkit-box;
    flex: none;
    overflow: hidden;
    -webkit-box-orient: vertical;
    -webkit-line-clamp: 5;
    white-space: pre-line;
}

.answered .question,
.dead .question {
    -webkit-line-clamp: 3;
}

.answered.dead .question,
.answered.dated .question {
    -webkit-line-clamp: 2;
}

.until {
    flex: none;
    font-size: 0.8125rem;
}

.tag {
    flex: none;
    align-self: start;
    padding: 0 8px;
    background: #fff;
    font-size: 0.875rem;
}

.answer {
    z-index: 1;
    flex: none;
    margin: auto -2px 4px 10px;
    padding: 8px 10px;
    background: var(--answer);
    box-shadow: 0 1px 0 #0002, 0 7px 8px -5px rgb(30 30 28 / 0.56);
    font: var(--hand);
    rotate: 1.4deg;
}

.answer span {
    -webkit-line-clamp: 2;
}

/* 束の中で下になった付箋 */
.covered {
    height: var(--strip);
    box-shadow: 0 -1px 0 rgb(30 30 28 / 0.25);
}

.covered::before {
    display: none;
}

.covered button {
    flex-direction: row;
    align-items: center;
    padding-block: 0;
}

.covered .question {
    flex: 1;
    -webkit-line-clamp: 1;
}

.covered .until {
    display: none;
}

/* 答えた付箋は、ピンクの端だけを見せる */
.covered .answer {
    align-self: stretch;
    width: 26px;
    margin: 8px -20px 8px 0;
    padding: 0;
    overflow: hidden;
    color: transparent;
}

@media (max-width: 860px) {
    button {
        padding-inline: 10px;
        font-size: 0.9375rem;
    }
}
</style>

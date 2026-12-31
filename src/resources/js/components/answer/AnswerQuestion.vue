<script setup>
// 回答ページの質問 1 つ：一覧の行と、押すと下に開く回答の欄。もう答えられない質問は、理由と書いた答えだけを出す
import { computed, nextTick, onUnmounted, ref, watch } from 'vue';
import { answerText, isUnknown, stateOf, whyText } from '../../composables/useAnswers';
import { formatDeadline } from '../../utils/datetime';
import StatusBadge from '../ui/StatusBadge.vue';
import UiIcon from '../ui/UiIcon.vue';

const props = defineProps({
    question: { type: Object, required: true },
    opened: { type: Boolean, required: true },
    // 期限が近いので、目立たせる
    soon: { type: Boolean, required: true },
    // 何も答えずに「送信」を押したときの、注意の文を出すか
    asking: { type: Boolean, required: true },
    disabled: { type: Boolean, required: true },
});
const emit = defineEmits(['toggle', 'write']);

const state = computed(() => stateOf(props.question));
const answerable = computed(() => ['todo', 'draft'].includes(state.value));
// 行には質問文の 1 行目を出し、残りは開いた中に出す
const lines = computed(() => props.question.body.trim().split('\n'));
const rest = computed(() => lines.value.slice(1).join('\n').trim());
// 開いた中に出す物があるか。もう答えられない 1 行の質問に、何も書いていなければ無い
const hasPanel = computed(() => answerable.value || Boolean(rest.value || props.question.sent || answerText(props.question)));
const field = computed(() => (props.question.options.length ? 'その他・補足' : 'ご回答'));

const formEl = ref(null);
const textEl = ref(null);

// 欄を、書いた分だけ縦に伸ばす。画面の幅が変わったとき（スマホを横にしたときなど）も合わせ直す。
// 高さを測る間は欄が 1 行に縮む。ページの終わり近くでは、その間に画面の位置がずれるので、元に戻す
function grow() {
    const el = textEl.value;
    if (el) {
        const { scrollX, scrollY } = window;
        el.style.height = 'auto';
        el.style.height = `${el.scrollHeight}px`;
        window.scrollTo(scrollX, scrollY);
    }
}
const observer = new ResizeObserver(grow);
watch(textEl, (el) => {
    observer.disconnect();
    if (el) {
        // 監視の最初の知らせは後から届く。親が欄の高さを測る前に（AnswerList の showPanel）、先に伸ばしておく
        grow();
        observer.observe(el);
    }
}, { flush: 'post' });
onUnmounted(() => observer.disconnect());

function onInput(event) {
    emit('write', { text: event.target.value });
    grow();
}

// 続けて押した 2 回目（detail が 2 以上）は受け付けない。選択肢を 2 回押すと、1 回目で出てきたこのボタンに 2 回目が当たるため
async function clear(event) {
    if (event.detail > 1) {
        return;
    }
    emit('write', { optionId: null });
    await nextTick();
    formEl.value.querySelector('input').focus();
}
</script>

<template>
    <li>
        <h3>
            <button
                :id="`answer-row-${question.id}`"
                type="button"
                class="grid w-full cursor-pointer grid-cols-[auto_minmax(0,1fr)] gap-x-4 gap-y-1 px-4 py-3 text-left hover:bg-gray-50 focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-blue-600 sm:grid-cols-[5.5rem_minmax(0,1fr)_auto]"
                :class="{ 'bg-gray-50': opened && hasPanel }"
                :aria-expanded="hasPanel ? opened : undefined"
                :aria-controls="hasPanel ? `answer-panel-${question.id}` : undefined"
                @click="emit('toggle', $event)"
            >
                <span><StatusBadge
                    kind="answer"
                    :value="state"
                /></span>
                <span class="font-medium leading-snug max-sm:col-span-2 max-sm:row-start-2 sm:pt-0.5">
                    {{ lines[0] }}
                    <span
                        v-if="question.err"
                        class="mt-1 block text-sm font-normal"
                        :class="state === 'done' ? 'text-gray-600' : 'text-red-700'"
                    >{{ whyText(question) }}</span>
                </span>
                <span
                    v-if="answerable"
                    class="text-right text-sm"
                    :class="soon ? 'font-medium text-amber-900' : 'text-gray-600'"
                >{{ formatDeadline(question.expiresAt) }} まで</span>
            </button>
        </h3>

        <div
            v-if="opened && hasPanel"
            :id="`answer-panel-${question.id}`"
            class="space-y-4 border-t border-gray-100 px-4 pb-5 pt-4 sm:pl-30 sm:pr-5"
        >
            <p
                v-if="rest"
                class="whitespace-pre-line"
            >
                {{ rest }}
            </p>

            <fieldset
                v-if="answerable"
                ref="formEl"
                class="space-y-3"
                :disabled="disabled"
            >
                <legend class="sr-only">
                    {{ lines[0] }}
                </legend>
                <ul v-if="question.options.length">
                    <li
                        v-for="(option, index) in question.options"
                        :key="option.id"
                        class="flex min-h-10 items-center gap-4"
                    >
                        <label class="-mx-2 flex flex-1 cursor-pointer gap-2.5 rounded px-2 py-2 hover:bg-gray-50">
                            <input
                                type="radio"
                                class="mt-1 size-4.5 shrink-0"
                                :name="`answer-${question.id}`"
                                :checked="question.optionId === option.id"
                                @change="emit('write', { optionId: option.id })"
                            >
                            <span class="min-w-0">{{ option.body }}</span>
                        </label>
                        <button
                            v-if="index === question.options.length - 1 && question.optionId !== null"
                            type="button"
                            class="min-h-9 shrink-0 cursor-pointer rounded bg-white px-3 text-sm ring-1 ring-inset ring-gray-300 hover:bg-gray-50 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-blue-600"
                            @click="clear"
                        >
                            選択を解除
                        </button>
                    </li>
                </ul>
                <div>
                    <label
                        :for="`answer-text-${question.id}`"
                        class="text-sm font-semibold"
                    >{{ field }}</label>
                    <textarea
                        :id="`answer-text-${question.id}`"
                        ref="textEl"
                        rows="1"
                        maxlength="10000"
                        autocomplete="off"
                        class="mt-1 block w-full resize-none overflow-hidden rounded border-0 bg-white px-3 py-2 ring-1 ring-inset ring-gray-300 focus:ring-2 focus:ring-blue-600"
                        :value="question.text"
                        @input="onInput"
                    />
                </div>
                <p
                    v-if="asking && state === 'todo'"
                    class="text-sm text-red-700"
                    role="alert"
                >
                    {{ question.options.length ? `選択肢を選ぶか、「${field}」に入力してください。` : `「${field}」に入力してください。` }}
                </p>
            </fieldset>

            <template v-else-if="question.sent">
                <ul
                    v-if="question.options.length"
                    class="space-y-1"
                    aria-label="選択肢"
                >
                    <li
                        v-for="option in question.options"
                        :key="option.id"
                        class="-mx-2 flex items-center gap-2 rounded px-2 py-1.5"
                        :class="{ 'bg-green-50 font-medium ring-1 ring-inset ring-green-300': option.label === question.sent.option_label }"
                    >
                        <span class="min-w-0">{{ option.body }}</span>
                        <span
                            v-if="option.label === question.sent.option_label"
                            class="text-green-800"
                        ><UiIcon name="check" /><span class="sr-only">選んだ回答</span></span>
                    </li>
                </ul>
                <div v-if="question.sent.body">
                    <p class="text-sm font-semibold">
                        {{ field }}
                    </p>
                    <p class="mt-1 whitespace-pre-line">
                        {{ question.sent.body }}
                    </p>
                </div>
            </template>

            <!-- もう答えられない質問。書いた答えは、控えられるように残す -->
            <div v-else-if="answerText(question)">
                <p class="text-sm font-semibold">
                    {{ isUnknown(question) ? '入力した内容' : '送信されていない内容' }}
                </p>
                <p class="mt-1 whitespace-pre-line">
                    {{ answerText(question) }}
                </p>
            </div>
        </div>
    </li>
</template>

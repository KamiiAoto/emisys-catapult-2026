<script setup>
// お客様用の回答ページの URL をコピーするボタン（#232・API 仕様 5-3 の answer_url）。URL はプロジェクトに 1 つで、いつ見ても同じ。
// どのタブからでもコピーできるように、プロジェクトの名前の横に置く（ProjectHeader）。
// URL の文字は、ふだんは出さない。コピーできなかったときだけ、自分で選んでコピーできるように、欄に出す
import { nextTick, ref, watch } from 'vue';
import { useCopy } from '../../composables/useCopy';
import BaseButton from '../ui/BaseButton.vue';
import UiIcon from '../ui/UiIcon.vue';

const props = defineProps({
    // サーバで読めなくなったときは ""（5-3）
    url: { type: String, required: true },
});

const inputEl = ref(null);
const { state, copy, reset } = useCopy();

// 別の URL に変わったら、前の「コピーしました」を消す
watch(() => props.url, reset);

// 欄を押したら全部選ぶ。既定の動き（押した所にカーソルを置く）は止める（WebKit では、選んだ範囲が外れるため）
function selectAll() {
    inputEl.value?.focus();
    inputEl.value?.select();
}

async function copyUrl() {
    await copy(props.url);
    if (state.value === 'failed') {
        // 選んだ状態にして、そのままキーでコピーできるようにする
        await nextTick();
        selectAll();
    }
}
</script>

<template>
    <div class="md:flex md:flex-col md:items-end">
        <!-- 「コピーしました」に変わっても、幅が変わらないようにする -->
        <BaseButton
            v-if="url"
            variant="secondary"
            class="min-w-61"
            @click="copyUrl"
        >
            <UiIcon :name="state === 'done' ? 'check' : 'copy'" />
            {{ state === 'done' ? 'コピーしました' : '回答ページの URL をコピー' }}
        </BaseButton>
        <p
            v-else
            class="text-sm text-red-700"
        >
            お客様用の回答ページの URL を表示できません。作り直しが必要です。
        </p>
        <div
            v-if="url && state === 'failed'"
            class="mt-2 md:w-72 lg:w-88"
        >
            <p
                class="text-sm text-red-700"
                role="alert"
            >
                コピーできませんでした。URL を選んでコピーしてください。
            </p>
            <input
                id="answer-link"
                ref="inputEl"
                :value="url"
                readonly
                aria-label="お客様用の回答ページの URL"
                class="mt-1.5 block w-full rounded border-0 bg-white px-3 py-2 font-mono text-sm ring-1 ring-inset ring-gray-300 focus:ring-2 focus:ring-blue-600"
                @focus="$event.target.select()"
                @mousedown.prevent="selectAll"
            >
        </div>
        <span
            class="sr-only"
            role="status"
        >{{ state === 'done' ? 'コピーしました' : '' }}</span>
    </div>
</template>

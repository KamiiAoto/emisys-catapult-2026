<script setup>
// お客様用の回答ページの URL と、コピーのボタン（#232・API 仕様 5-3 の answer_url）。URL はプロジェクトに 1 つで、いつ見ても同じ
import { ref, watch } from 'vue';
import BaseButton from '../ui/BaseButton.vue';

const props = defineProps({
    // サーバで読めなくなったときは ""（5-3）
    url: { type: String, required: true },
});

const inputEl = ref(null);
const copied = ref(false);
const failed = ref(false);

// 別の URL に変わったら、前の「コピーしました」を消す
watch(() => props.url, () => {
    copied.value = false;
    failed.value = false;
});

// 欄を押したら全部選ぶ。既定の動き（押した所にカーソルを置く）は止める（WebKit では、選んだ範囲が外れるため）
function selectAll() {
    inputEl.value.focus();
    inputEl.value.select();
}

async function copy() {
    const url = props.url;
    copied.value = false;
    failed.value = false;
    let ok = true;
    try {
        await navigator.clipboard.writeText(url);
    } catch {
        ok = false;
    }
    // 待っている間に別の URL に変わっていたら、結果を出さない
    if (url !== props.url) {
        return;
    }
    copied.value = ok;
    failed.value = !ok;
    if (!ok) {
        // 選んだ状態にして、そのままキーでコピーできるようにする
        inputEl.value?.focus();
    }
}
</script>

<template>
    <div class="space-y-2 rounded bg-white p-4 ring-1 ring-gray-200">
        <h2
            id="answer-link-title"
            class="text-base font-semibold"
        >
            お客様用の回答ページ
        </h2>
        <div
            v-if="url"
            class="flex items-center gap-2"
        >
            <input
                id="answer-link"
                ref="inputEl"
                :value="url"
                readonly
                aria-labelledby="answer-link-title"
                class="block min-w-0 flex-1 rounded border-0 px-3 py-2 font-mono text-sm ring-1 ring-inset ring-gray-300 focus:ring-2 focus:ring-blue-600"
                @focus="$event.target.select()"
                @mousedown.prevent="selectAll"
            >
            <BaseButton
                variant="secondary"
                class="shrink-0"
                @click="copy"
            >
                {{ copied ? '✓ コピーしました' : 'コピー' }}
            </BaseButton>
        </div>
        <p
            v-else
            class="text-sm text-red-700"
        >
            URL を表示できません。作り直しが必要です。
        </p>
        <p
            v-if="failed"
            class="text-sm text-red-700"
            role="alert"
        >
            コピーできませんでした。URL を選んでコピーしてください。
        </p>
    </div>
</template>

<script setup>
// まだ作っていない画面の仮の中身。画面の名前・作る Issue・使う API と、その API が返した JSON を出す。
// 各画面の Issue（F1〜F6）で、この部品を消して本当の中身に置き換える。
import { computed } from 'vue';
import { useApiGet } from '../composables/useApiGet';

const props = defineProps({
    title: { type: String, required: true },
    issue: { type: String, required: true },
    // 例：'/api/projects'。空なら API を呼ばない
    apiPath: { type: String, default: '' },
});

const { data, error, loading } = useApiGet(() => props.apiPath);

const json = computed(() => (data.value ? JSON.stringify(data.value, null, 2) : ''));
</script>

<template>
    <section class="space-y-4">
        <h1 class="text-2xl font-semibold">
            {{ title }}
        </h1>
        <p class="text-sm text-gray-600">
            この画面は {{ issue }} で作ります（今は仮の中身）。
        </p>
        <template v-if="apiPath">
            <p class="text-sm">
                使う API：<code class="rounded bg-gray-100 px-1">GET {{ apiPath }}</code>
            </p>
            <p
                v-if="loading"
                class="text-sm text-gray-500"
            >
                読み込んでいます…
            </p>
            <p
                v-else-if="error"
                class="text-sm text-red-700"
                role="alert"
            >
                読み込めませんでした：{{ error.message }}
            </p>
            <pre
                v-else
                class="max-h-[60vh] overflow-auto rounded bg-gray-900 p-4 text-xs text-gray-100"
            >{{ json }}</pre>
        </template>
    </section>
</template>

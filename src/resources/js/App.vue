<script setup>
import { ref } from 'vue';

// 動作確認用のサンプル。画面ができたら置き換える
const count = ref(0);
</script>

<template>
    <main class="min-h-screen flex flex-col items-center justify-center gap-4">
        <h1 class="text-2xl font-semibold">
            emisys-catapult-2026
        </h1>
        <p>Laravel + Vue が動いています。</p>
        <button
            class="rounded bg-blue-600 px-4 py-2 text-white hover:bg-blue-700"
            @click="count++"
        >
            クリック: {{ count }}
        </button>
    </main>
</template>

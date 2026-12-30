<script setup>
// お客様の回答ページの枠：上の帯（アプリの名前だけ）＋中身。開発者の画面（AppLayout）と見た目をそろえる。
// 名前は、環境ごとに変わる VITE_APP_NAME を使わず、ログイン画面と同じく固定する
import DevPageLinks from '../components/DevPageLinks.vue';
</script>

<template>
    <div class="min-h-screen bg-gray-50 text-gray-900">
        <header class="bg-primary">
            <p class="mx-auto max-w-6xl px-4 py-3 text-lg font-semibold text-white">
                karitore
            </p>
        </header>
        <main class="mx-auto max-w-6xl px-4 py-6">
            <slot />
        </main>
        <DevPageLinks />
    </div>
</template>

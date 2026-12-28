<script setup>
// 帯の無い枠。ログイン画面と、ページが見つからない画面で使う（どちらも CodeScene.vue が画面いっぱいに広がる）。
import DevPageLinks from '../components/DevPageLinks.vue';
</script>

<template>
    <div class="min-h-screen bg-gray-50 text-gray-900">
        <main>
            <slot />
        </main>
        <DevPageLinks />
    </div>
</template>

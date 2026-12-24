<script setup>
// 帯の無い枠。ログイン画面と、ページが見つからない画面で使う。
import DevPageLinks from '../components/DevPageLinks.vue';
</script>

<template>
    <div class="min-h-screen bg-gray-50 text-gray-900">
        <main class="mx-auto max-w-2xl px-4 py-10">
            <slot />
        </main>
        <DevPageLinks />
    </div>
</template>

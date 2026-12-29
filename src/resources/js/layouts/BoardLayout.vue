<script setup>
// 画面の幅いっぱいを使う枠。お客様の回答ページ（付箋のボード）で使う。
import DevPageLinks from '../components/DevPageLinks.vue';
</script>

<template>
    <main>
        <slot />
    </main>
    <DevPageLinks />
</template>

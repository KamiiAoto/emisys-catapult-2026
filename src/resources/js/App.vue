<script setup>
import { computed } from 'vue';
import { useRoute } from 'vue-router';
import AppLayout from './layouts/AppLayout.vue';
import PlainLayout from './layouts/PlainLayout.vue';

// 画面ごとの枠（router.js の meta.layout）を選ぶ
const route = useRoute();
const layout = computed(() => (route.meta.layout === 'plain' ? PlainLayout : AppLayout));
</script>

<template>
    <component :is="layout">
        <RouterView />
    </component>
</template>

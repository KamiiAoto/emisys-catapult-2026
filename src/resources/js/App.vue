<script setup>
import { computed } from 'vue';
import { useRoute } from 'vue-router';
import ConfirmDialog from './components/ui/ConfirmDialog.vue';
import AppLayout from './layouts/AppLayout.vue';
import CustomerLayout from './layouts/CustomerLayout.vue';
import PlainLayout from './layouts/PlainLayout.vue';

// 画面ごとの枠（router.js の meta.layout）を選ぶ
const route = useRoute();
const LAYOUTS = { plain: PlainLayout, customer: CustomerLayout };
const layout = computed(() => LAYOUTS[route.meta.layout] ?? AppLayout);
</script>

<template>
    <component :is="layout">
        <RouterView />
    </component>
    <ConfirmDialog />
</template>

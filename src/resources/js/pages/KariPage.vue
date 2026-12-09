<script setup>
// 仮置き詳細と質問作成（F4 #17）。今は仮の中身
import { useRoute } from 'vue-router';
import PagePlaceholder from '../components/PagePlaceholder.vue';

const route = useRoute();
</script>

<template>
    <PagePlaceholder
        title="仮置き詳細"
        issue="F4（#17）"
        :api-path="`/api/karis/${route.params.kari}`"
    />
</template>

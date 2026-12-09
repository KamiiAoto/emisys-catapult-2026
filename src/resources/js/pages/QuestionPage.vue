<script setup>
// 質問詳細（F5 #18）。今は仮の中身
import { useRoute } from 'vue-router';
import PagePlaceholder from '../components/PagePlaceholder.vue';

const route = useRoute();
</script>

<template>
    <PagePlaceholder
        title="質問詳細"
        issue="F5（#18）"
        :api-path="`/api/questions/${route.params.question}`"
    />
</template>

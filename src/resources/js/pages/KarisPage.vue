<script setup>
// 仮置き一覧（F3 #16）。今は仮の中身
import { useRoute } from 'vue-router';
import PagePlaceholder from '../components/PagePlaceholder.vue';

const route = useRoute();
</script>

<template>
    <PagePlaceholder
        title="仮置き一覧"
        issue="F3（#16）"
        :api-path="`/api/projects/${route.params.project}/karis`"
    />
</template>

<script setup>
// お客様の回答フォーム（F6 #19）。ログインしない人が見る。今は仮の中身
import { useRoute } from 'vue-router';
import PagePlaceholder from '../components/PagePlaceholder.vue';

const route = useRoute();
</script>

<template>
    <PagePlaceholder
        title="ご回答のお願い"
        issue="F6（#19）"
        :api-path="`/api/answer/${route.params.token}`"
    />
</template>

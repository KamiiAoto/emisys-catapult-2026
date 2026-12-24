<script setup>
// お客様の回答ページ（API 仕様 8章）。お客様はログインしないで、プロジェクトに 1 つのリンク（/answer/{token}）から開く。
import { useRoute } from 'vue-router';
import AnswerBoard from '../components/answer/AnswerBoard.vue';

const route = useRoute();
</script>

<template>
    <!-- key：別のリンクへ移ったら、前のリンクの付箋・お名前・送った結果をまとめて捨てる -->
    <AnswerBoard
        :key="route.params.token"
        :token="route.params.token"
    />
</template>

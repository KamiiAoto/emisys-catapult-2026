<script setup>
// お客様の回答ページ（API 仕様 8章）。お客様はログインしないで、プロジェクトに 1 つのリンク（/answer#文字）から開く。
// 「#」の後ろはサーバへ送られないので、リンクの文字がアクセスログに残らない（#244）
import { computed } from 'vue';
import { useRoute } from 'vue-router';
import AnswerBoard from '../components/answer/AnswerBoard.vue';

const route = useRoute();
const token = computed(() => route.hash.slice(1));
</script>

<template>
    <!-- key：別のリンクへ移ったら、前のリンクの付箋・お名前・送った結果をまとめて捨てる -->
    <AnswerBoard
        :key="token"
        :token="token"
    />
</template>

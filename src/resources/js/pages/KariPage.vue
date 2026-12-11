<script setup>
// 仮置き詳細（F4 #17）の画面。中身は components/karis/KariDetail.vue。
// 別の仮置きへ移ったら（/karis/1 → /karis/2）、中身の部品ごと作り直す（key）。
// 入力欄・エラーと、前の仮置きで送っていた物の返事を、次の仮置きへ持ち越さない（PR #73 のレビュー A・B）。
// 処理中の印だけは、仮置きごとに部品の外に持つ（composables/useKariPending.js）。A → B → A と戻っても、
// A で出した頼みが終わるまでは、同じ頼みを押せない（PR #73 のレビュー 1）
import { useRoute } from 'vue-router';
import KariDetail from '../components/karis/KariDetail.vue';

const route = useRoute();
</script>

<template>
    <KariDetail
        :key="route.params.kari"
        :kari-id="route.params.kari"
    />
</template>

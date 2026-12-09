<script setup>
// どの画面にも当たらない URL
import BaseButton from '../components/ui/BaseButton.vue';
</script>

<template>
    <section class="space-y-4 text-center">
        <h1 class="text-2xl font-semibold">
            ページが見つかりません
        </h1>
        <p class="text-sm text-gray-600">
            URL が間違っているか、ページが無くなりました。
        </p>
        <BaseButton to="/projects">
            プロジェクトの一覧へ
        </BaseButton>
    </section>
</template>

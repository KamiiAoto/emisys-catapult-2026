<script setup>
// どの画面にも当たらない URL（見た目は #257。ログイン画面と同じ絵を使う）
import CodeScene from '../components/login/CodeScene.vue';
import BaseButton from '../components/ui/BaseButton.vue';
</script>

<template>
    <CodeScene state="lost">
        <!-- 狭いときは「ページが」の後でだけ折り返す -->
        <h1 class="text-2xl font-semibold break-keep">
            ページが<wbr>見つかりません
        </h1>
        <BaseButton
            to="/projects"
            class="mt-7 min-h-12.5 w-full"
        >
            プロジェクトの一覧へ
        </BaseButton>
    </CodeScene>
</template>

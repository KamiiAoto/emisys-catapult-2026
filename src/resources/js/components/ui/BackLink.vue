<script setup>
// 画面の左上の「← …に戻る」のリンク。
// - 1つ前に見ていた画面が行き先と同じなら、ブラウザの「戻る」と同じ動きをする。
//   一覧の絞り込み（URL の ?status=… など）と、見ていた位置（router.js の scrollBehavior）がそのまま残る
// - 直接開いたときや、ほかの画面から来たときは、to へ普通に移る
// 例：<BackLink :to="{ name: 'projects.index' }">プロジェクト一覧に戻る</BackLink>
import { useRouter } from 'vue-router';
import UiIcon from './UiIcon.vue';

const props = defineProps({
    to: { type: [String, Object], required: true },
});

const router = useRouter();

// 1つ前の画面の URL（vue-router が履歴に残している）。行き先と違う画面なら null
function previous() {
    const back = router.options.history.state.back;
    return typeof back === 'string' && router.resolve(back).path === router.resolve(props.to).path ? back : null;
}

function go(event) {
    // 新しいタブで開く操作（Ctrl・⌘・Shift など）は、ブラウザに任せる
    if (event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) {
        return;
    }
    event.preventDefault();
    if (previous()) {
        router.back();
    } else {
        router.push(props.to);
    }
}
</script>

<template>
    <a
        :href="router.resolve(previous() ?? to).href"
        class="inline-flex items-center gap-1 text-sm text-gray-600 hover:text-gray-900 hover:underline"
        @click="go"
    >
        <UiIcon name="back" />
        <slot />
    </a>
</template>

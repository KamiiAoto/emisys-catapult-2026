<script setup>
// 開発中（npm run dev）だけ、画面の下に全部の画面へのリンクを出す。
// 画面がまだつながっていなくても、どの画面にも移れるようにするため。番号は例の JSON にある ID。
const isDev = import.meta.env.DEV;

const links = [
    { to: '/login', label: 'ログイン（F1）' },
    { to: '/projects', label: 'プロジェクト（F2）' },
    { to: '/projects/1', label: 'プロジェクトの詳細（F2）' },
    { to: '/projects/1/karis', label: '仮置き一覧（F3）' },
    { to: '/karis/1', label: '仮置き詳細（F4）' },
    { to: '/questions/1', label: '質問詳細（F5）' },
    { to: '/answer/3f9a1c7e5b2d4a8f9c0e1b2a3d4c5e6f', label: '回答フォーム（F6）' },
    { to: '/ui', label: '共通の部品（F0）' },
];
</script>

<template>
    <footer
        v-if="isDev"
        class="mx-auto max-w-6xl border-t border-dashed border-gray-300 px-4 py-4 text-xs text-gray-600"
    >
        <p class="mb-2 font-medium">
            画面の一覧（開発中だけ出る）
        </p>
        <ul class="flex flex-wrap gap-x-4 gap-y-1">
            <li
                v-for="link in links"
                :key="link.to"
            >
                <RouterLink
                    :to="link.to"
                    class="underline hover:text-gray-900"
                >
                    {{ link.label }}
                </RouterLink>
            </li>
        </ul>
    </footer>
</template>

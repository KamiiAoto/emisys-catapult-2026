<script setup>
// 開発者の画面の枠：上の帯（アプリの名前・メニュー・ログイン中の人・ログアウト）＋中身。
// ログインしていないときにログイン画面へ戻すのは router.js（F1 #14）。
import { ref } from 'vue';
import { useRouter } from 'vue-router';
import { forgetMe, me } from '../api/auth';
import { api, isMock } from '../api/client';
import BaseButton from '../components/ui/BaseButton.vue';
import DevPageLinks from '../components/DevPageLinks.vue';

const appName = import.meta.env.VITE_APP_NAME || 'emisys';
const router = useRouter();

const loggingOut = ref(false);
async function logout() {
    loggingOut.value = true;
    try {
        await api.post('/api/logout');
        forgetMe();
        router.push('/login');
    } finally {
        loggingOut.value = false;
    }
}
</script>

<template>
    <div class="min-h-screen bg-gray-50 text-gray-900">
        <header class="border-b border-gray-200 bg-white">
            <div class="mx-auto flex max-w-6xl items-center gap-6 px-4 py-3">
                <RouterLink
                    to="/projects"
                    class="text-lg font-semibold"
                >
                    {{ appName }}
                </RouterLink>
                <nav class="flex gap-4 text-sm">
                    <RouterLink
                        to="/projects"
                        class="text-gray-700 hover:text-gray-900"
                        active-class="font-semibold text-gray-900"
                    >
                        プロジェクト
                    </RouterLink>
                </nav>
                <div class="ml-auto flex items-center gap-3 text-sm">
                    <span
                        v-if="isMock"
                        class="rounded bg-amber-100 px-2 py-0.5 text-xs font-medium text-amber-900"
                        title="例の JSON を出しています。本物の API につなぐときは .env に VITE_API_MOCK=false"
                    >
                        モック
                    </span>
                    <span v-if="me">{{ me.name }}</span>
                    <BaseButton
                        variant="secondary"
                        :loading="loggingOut"
                        @click="logout"
                    >
                        ログアウト
                    </BaseButton>
                </div>
            </div>
        </header>
        <main class="mx-auto max-w-6xl px-4 py-6">
            <slot />
        </main>
        <DevPageLinks />
    </div>
</template>

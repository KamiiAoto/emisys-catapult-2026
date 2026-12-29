<script setup>
// 開発者の画面の枠：上の帯（アプリの名前・メニュー・ログイン中の人・ログアウト）＋中身。
// ログインしていないときにログイン画面へ戻すのは router.js（F1 #14）。
import { ref } from 'vue';
import { useRouter } from 'vue-router';
import { ApiError } from '../api/ApiError';
import { forgetMe, me } from '../api/auth';
import { api, isMock } from '../api/client';
import BaseButton from '../components/ui/BaseButton.vue';
import DevPageLinks from '../components/DevPageLinks.vue';
import NoticeList from '../components/ui/NoticeList.vue';

const appName = import.meta.env.VITE_APP_NAME || 'emisys';
const router = useRouter();

const loggingOut = ref(false);
const logoutFailed = ref(false);
async function logout() {
    loggingOut.value = true;
    logoutFailed.value = false;
    try {
        await api.post('/api/logout');
    } catch (e) {
        // 401＝もうログインしていない。ログアウトできたのと同じに扱う
        if (!(e instanceof ApiError && e.status === 401)) {
            // 419・500 など。ログインがまだ残っているかもしれないので、ログイン画面へは移さない（#68 のレビュー）
            logoutFailed.value = true;
            return;
        }
    } finally {
        loggingOut.value = false;
    }
    forgetMe();
    router.push('/login');
}
</script>

<template>
    <div class="min-h-screen bg-gray-50 text-gray-900">
        <header class="bg-primary text-gray-100">
            <div class="mx-auto flex max-w-6xl items-center gap-6 px-4 py-3">
                <RouterLink
                    to="/projects"
                    class="shrink-0 text-lg font-semibold text-white"
                >
                    {{ appName }}
                </RouterLink>
                <!-- スマホの幅では出さない（左の名前を押すと、同じ画面へ移れる） -->
                <nav class="hidden shrink-0 gap-4 text-sm sm:flex">
                    <RouterLink
                        to="/projects"
                        class="text-gray-100 hover:text-white"
                        active-class="font-semibold text-white"
                    >
                        プロジェクト
                    </RouterLink>
                </nav>
                <div class="ml-auto flex min-w-0 items-center gap-3 text-sm">
                    <span
                        v-if="isMock"
                        class="shrink-0 rounded bg-amber-100 px-2 py-0.5 text-xs font-medium text-amber-900"
                        title="例の JSON を出しています。本物の API につなぐときは .env の VITE_API_MOCK を false にする"
                    >
                        モック
                    </span>
                    <span
                        v-if="me"
                        class="truncate"
                    >{{ me.name }}</span>
                    <BaseButton
                        variant="inverse"
                        class="shrink-0"
                        :loading="loggingOut"
                        @click="logout"
                    >
                        ログアウト
                    </BaseButton>
                </div>
            </div>
            <p
                v-if="logoutFailed"
                class="mx-auto max-w-6xl px-4 pb-3 text-right text-sm text-red-200"
                role="alert"
            >
                ログアウトできませんでした。もう一度押してください。
            </p>
        </header>
        <main class="mx-auto max-w-6xl px-4 py-6">
            <slot />
        </main>
        <DevPageLinks />
        <NoticeList />
    </div>
</template>

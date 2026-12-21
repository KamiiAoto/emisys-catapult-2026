<script setup>
// ログイン（F1 #14・API 仕様 4章）。ログインは GitHub だけ（メールとパスワードの欄・新規登録の画面は作らない）。
// - 「GitHub でログイン」は /auth/github へ移るリンク（API を呼ぶのではなく、ページごと移る）。
//   GitHub で許可すると、サーバがプロジェクト一覧（/projects）へ移す（4-2）。
// - 失敗したとき・許可しなかったときは、サーバが /login?error=github へ戻す。
// - モックのときは /auth/github がまだ無いので、押すとログインした状態にして、プロジェクト一覧へ移る。
import { computed } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { isMock } from '../api/client';
import { mockLogin } from '../api/mock';
import BaseButton from '../components/ui/BaseButton.vue';

const appName = import.meta.env.VITE_APP_NAME || 'emisys';
const route = useRoute();
const router = useRouter();

const failed = computed(() => route.query.error === 'github');

function loginWithMock() {
    mockLogin();
    router.push('/projects');
}
</script>

<template>
    <section class="mx-auto max-w-sm space-y-6 rounded-lg bg-white p-8 text-center shadow-sm ring-1 ring-gray-200">
        <div class="space-y-2">
            <p class="text-sm font-semibold text-gray-500">
                {{ appName }}
            </p>
            <h1 class="text-2xl font-semibold">
                ログイン
            </h1>
            <p class="text-sm text-gray-600">
                GitHub のアカウントでログインします。
            </p>
        </div>

        <p
            v-if="failed"
            class="rounded bg-red-50 px-3 py-2 text-sm text-red-800 ring-1 ring-inset ring-red-300"
            role="alert"
        >
            GitHub でログインできませんでした。<br>
            もう一度お試しください。
        </p>

        <BaseButton
            v-if="isMock"
            class="w-full"
            @click="loginWithMock"
        >
            GitHub でログイン
        </BaseButton>
        <BaseButton
            v-else
            href="/auth/github"
            class="w-full"
        >
            GitHub でログイン
        </BaseButton>

        <p
            v-if="isMock"
            class="text-xs text-gray-500"
        >
            モック：押すと、ログインした状態でプロジェクト一覧へ移ります（GitHub へは移りません）。
        </p>
    </section>
</template>

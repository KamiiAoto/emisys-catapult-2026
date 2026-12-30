<script setup>
// ログイン（F1 #14・見た目は #257・API 仕様 4章）。ログインは GitHub だけ（メールとパスワードの欄・新規登録の画面は作らない）。
// - 「GitHub でログイン」は /auth/github へ移るリンク（API を呼ぶのではなく、ページごと移る）。
//   GitHub で許可すると、サーバがプロジェクト一覧（/projects）へ移す（4-2）。
// - 失敗したとき・許可しなかったときは、サーバが /login?error=github へ戻す。
// - モックのときは /auth/github がまだ無いので、押すとログインした状態にして、プロジェクト一覧へ移る。
import { computed, onBeforeUnmount, onMounted, ref, useTemplateRef } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { isMock } from '../api/client';
import { mockLogin } from '../api/mock';
import CodeScene from '../components/login/CodeScene.vue';
import BaseButton from '../components/ui/BaseButton.vue';

const route = useRoute();
const router = useRouter();

const leaving = ref(false);
const failed = computed(() => route.query.error === 'github' && !leaving.value);
const state = computed(() => {
    if (leaving.value) {
        return 'busy';
    }
    return failed.value ? 'failed' : 'idle';
});

const button = useTemplateRef('button');
const alert = useTemplateRef('alert');

let timer = null;
let leftAt = 0;
function stay() {
    clearTimeout(timer);
    leaving.value = false;
}
/** GitHub へ移るのを待つ間の見た目にする。移るのはリンクに任せる（動きが終わるのを待たせない） */
function leave(event) {
    // 新しいタブで開くときは、この画面は移らない
    if (event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) {
        return;
    }
    // 続けて押して 2 回送ると、GitHub から戻ったときの確かめ（state）が合わなくなることがある。
    // 読み込みを途中でやめた人が押し直せるように、止めるのは 3 秒だけ（やめたことは、画面からは分からない）
    if (leaving.value && Date.now() - leftAt < 3000) {
        event.preventDefault();
        return;
    }
    leaving.value = true;
    leftAt = Date.now();
    // 読み込みを途中でやめたときに、移動中の見た目のままにしない
    clearTimeout(timer);
    timer = setTimeout(stay, 15000);
}
// GitHub の画面から「戻る」で来ると、移る前の見た目のまま出ることがある（bfcache）
function onPageShow(event) {
    if (event.persisted) {
        stay();
    }
}
onMounted(() => window.addEventListener('pageshow', onPageShow));
onBeforeUnmount(() => {
    window.removeEventListener('pageshow', onPageShow);
    clearTimeout(timer);
});

function loginWithMock() {
    mockLogin();
    router.push('/projects');
}
</script>

<template>
    <CodeScene
        :state="state"
        :goal="button"
        :alert="alert"
    >
        <!-- VITE_APP_NAME は環境ごとに違う（手元は .env の APP_NAME、公開先は emisys-catapult-2026）ので、ここでは使わない -->
        <p class="name">
            karitore
        </p>
        <h1 class="mt-1.5 text-base font-medium text-gray-600">
            ログイン
        </h1>

        <p
            v-if="failed"
            ref="alert"
            class="mt-5 rounded bg-red-50 px-3.5 py-2.5 text-sm text-red-800 ring-1 ring-inset ring-red-300"
            role="alert"
        >
            GitHub でログインできませんでした。もう一度お試しください。
        </p>

        <div
            ref="button"
            class="mt-7"
        >
            <BaseButton
                :href="isMock ? null : '/auth/github'"
                class="go"
                :class="{ leaving }"
                @click="isMock ? loginWithMock() : leave($event)"
            >
                <svg
                    viewBox="0 0 16 16"
                    class="size-5 shrink-0 fill-current"
                    aria-hidden="true"
                >
                    <path d="M8 0C3.58 0 0 3.58 0 8c0 3.54 2.29 6.53 5.47 7.59.4.07.55-.17.55-.38 0-.19-.01-.82-.01-1.49-2.01.37-2.53-.49-2.69-.94-.09-.23-.48-.94-.82-1.13-.28-.15-.68-.52-.01-.53.63-.01 1.08.58 1.23.82.72 1.21 1.87.87 2.33.66.07-.52.28-.87.51-1.07-1.78-.2-3.64-.89-3.64-3.95 0-.87.31-1.59.82-2.15-.08-.2-.36-1.02.08-2.12 0 0 .67-.21 2.2.82.64-.18 1.32-.27 2-.27s1.36.09 2 .27c1.53-1.04 2.2-.82 2.2-.82.44 1.1.16 1.92.08 2.12.51.56.82 1.27.82 2.15 0 3.07-1.87 3.75-3.65 3.95.29.25.54.73.54 1.48 0 1.07-.01 1.93-.01 2.2 0 .21.15.46.55.38A8.01 8.01 0 0 0 16 8c0-4.42-3.58-8-8-8z" />
                </svg>
                {{ leaving ? 'GitHub へ移動中…' : 'GitHub でログイン' }}
            </BaseButton>
        </div>
        <!-- 読み上げ用。role="status" をボタンの中に置くと、ボタンの名前が読まれなくなる -->
        <p
            class="sr-only"
            role="status"
        >
            {{ leaving ? 'GitHub へ移動中…' : '' }}
        </p>

        <p
            v-if="isMock"
            class="mt-3 text-xs text-gray-500"
        >
            モック：押すと、ログインした状態でプロジェクト一覧へ移ります（GitHub へは移りません）。
        </p>
    </CodeScene>
</template>

<style scoped>
.name {
    font-size: clamp(36px, 4.4vw, 52px);
    font-weight: 600;
    letter-spacing: -0.02em;
    line-height: 1.1;
}

.go {
    width: 100%;
    min-height: 50px;
    font-size: 1rem;
}

.go.leaving {
    background: var(--color-gray-600);
}
</style>

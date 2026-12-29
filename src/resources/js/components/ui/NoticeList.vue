<script setup>
// 画面を離れた後の失敗の知らせ（composables/useNotice.js）。どこまで下に動かしていても見えるように、画面の上に重ねて出す
import { useRoute, useRouter } from 'vue-router';
import { closeNotice, notices } from '../../composables/useNotice';
import UiIcon from './UiIcon.vue';

const route = useRoute();
const router = useRouter();
// もうその画面にいるときは、リンクを出さない
function isHere(to) {
    return router.resolve(to).path === route.path;
}
</script>

<template>
    <div
        class="pointer-events-none fixed inset-x-4 top-4 z-20 flex flex-col items-end gap-2"
        role="alert"
    >
        <div
            v-for="notice in notices"
            :key="notice.key"
            class="pointer-events-auto flex w-full max-w-md items-start gap-2 rounded-md bg-red-50 py-3 pl-4 pr-2 text-sm text-red-900 shadow-card ring-1 ring-red-300"
        >
            <UiIcon
                name="warning"
                class="mt-0.5"
            />
            <div class="min-w-0 flex-1 wrap-anywhere">
                <p class="line-clamp-2 font-semibold">
                    {{ notice.title }}
                </p>
                <p class="mt-0.5">
                    {{ notice.text }}
                </p>
                <RouterLink
                    v-if="!isHere(notice.to)"
                    :to="notice.to"
                    class="mt-1 inline-block font-medium underline"
                    @click="closeNotice(notice.key)"
                >
                    {{ notice.link }}
                </RouterLink>
            </div>
            <button
                type="button"
                class="-my-1.5 inline-flex size-9 shrink-0 items-center justify-center rounded hover:bg-red-100 focus-visible:outline-2 focus-visible:outline-blue-600"
                aria-label="知らせを閉じる"
                @click="closeNotice(notice.key)"
            >
                <UiIcon name="close" />
            </button>
        </div>
    </div>
</template>
